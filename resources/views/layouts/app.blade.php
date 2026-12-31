<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" class="js" data-surface="{{ \App\Support\Ui\Surface::attribute() }}" data-pagination-label="{{ __('pagination.navigation') }}" @auth data-quick-flow="{{ ! empty($preferenceFrontendPayload['quickFlow'] ?? false) ? 'true' : 'false' }}" @endauth @if($isWorkspaceShell ?? false) data-workspace-shell="true" @endif @if(($isWorkspaceEmbed ?? false) && ! isset($exception)) data-workspace-embed="true" @endif @if(! (($isWorkspaceEmbed ?? false) && ! isset($exception)) && \App\Support\Ui\ShellChrome::enabled() && is_array($shellChromePayload ?? null)) data-shell-chrome="true" @endif @if(($isWorkspaceShell ?? false) || request()->attributes->get('locale.previewable_page')) data-locale-preview="true" @endif>

<head>
    @php
        $isWorkspaceEmbed = ($isWorkspaceEmbed ?? false) && ! isset($exception);
    @endphp
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="text-scale" content="scale">
    <meta name="color-scheme" content="light dark">
    <style>html[data-theme="dark"],html[data-theme="dark"] body{background-color:#14171B;color-scheme:dark;}</style>
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @auth
        <meta name="adasi-print-preview-url" content="{{ route('print-preview.show', ['printJob' => 'printjobplaceholder']) }}">
        <meta name="adasi-telemetry-enabled" content="{{ config('observability.frontend_telemetry_enabled', false) ? '1' : '0' }}">
        <meta name="adasi-telemetry-url" content="{{ route('telemetry.frontend.store') }}">
        @if(is_array($currentSessionMeta ?? null))
            <meta name="adasi-session-code" content="{{ $currentSessionMeta['code'] ?? '' }}">
            <meta name="adasi-session-route" content="{{ $currentSessionMeta['route'] ?? '' }}">
            <meta name="adasi-session-label" content="{{ $currentSessionMeta['label'] ?? '' }}">
            <meta name="adasi-session-module" content="{{ $currentSessionMeta['moduleKey'] ?? '' }}">
        @endif
    @endauth
    <script>
        window.AdasiLoginUrl = @js(route('login'));
        window.AdasiSession = @js(auth()->check() && (config('portal_session.cross_tab_logout') || config('portal_session.scoped_storage_cleanup')) ? [
            'crossTab' => (bool) config('portal_session.cross_tab_logout'),
            'cleanup' => (bool) config('portal_session.scoped_storage_cleanup'),
            'userId' => (int) auth()->id(),
            'statusUrl' => route('session.status'),
            'reconnectUrl' => route('session.reconnect'),
            'reauthUrl' => route('session.reauth'),
            'heartbeatUrl' => route('session.heartbeat'),
            'timing' => \App\Support\Auth\SessionLifecycle::remainingTimings(request()),
            'copy' => [
                'restored' => __('security.session_reconnect.restored'),
                'failed' => __('security.session_reconnect.failed'),
                'unauthenticated' => __('security.session_reconnect.unauthenticated'),
            ],
        ] : null);
    </script>
    <script>
        window.AdasiPortal = Object.assign(window.AdasiPortal || {}, {
            basePath: @js(\App\Support\PortalPath::baseUrl()),
            pathPrefix: @js(\App\Support\PortalPath::prefix()),
            httpPrefix: @js(\App\Support\PortalPath::httpPrefix()),
        });
    </script>
    <script>
        // Record navigation (First / Previous / Next / Last) paints the next record plain: no page fade.
        // The click leaves a short-lived marker; the next document consumes it before first paint.
        (() => {
            const KEY = 'adasi:skip-page-fade';
            const MAX_AGE_MS = 10000;
            try {
                const stamp = Number(sessionStorage.getItem(KEY));
                sessionStorage.removeItem(KEY);
                if (stamp > 0 && Date.now() - stamp < MAX_AGE_MS) {
                    document.documentElement.dataset.skipPageFade = 'true';
                }
            } catch (e) {}
            document.addEventListener('click', (event) => {
                if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                if (!(event.target instanceof Element) || !event.target.closest('a[data-record-nav]')) return;
                try { sessionStorage.setItem(KEY, String(Date.now())); } catch (e) {}
            }, true);
        })();
    </script>
    @if($workspaceShellEnabled ?? config('ui.workspace_shell.enabled', false))
        <script>
            (() => {
                const root = document.documentElement;
                if (@js($isWorkspaceShell ?? false)) {
                    root.dataset.workspaceShell = 'true';
                }
                if (@js($isWorkspaceEmbed ?? false)) {
                    root.dataset.workspaceEmbed = 'true';
                } else if (window.self !== window.top) {
                    try {
                        if (window.top.location && window.top.location.origin === window.location.origin) {
                            root.dataset.workspaceEmbed = 'true';
                        }
                    } catch (e) {}
                }
                window.AdasiWorkspaceShellConfig = @js($workspaceConfig ?? null);
            })();
        </script>
        @if(isset($workspaceConfig))
            <script id="adasi-workspace-shell-config" type="application/json">{!! json_encode($workspaceConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
        @endif
    @endif
    @auth
        <script>(()=>{const t=@js($preferenceFrontendPayload['theme'] ?? 'light');const e=t==='system'?(window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'):t;document.documentElement.dataset.theme=e;const m=document.querySelector?.('meta[name="color-scheme"]');if(m)m.setAttribute('content',e);})();</script>
    @endauth
    @if(!($isWorkspaceEmbed ?? false))
        @include('partials.auth-splash-bootstrap', ['authSplashLayout' => 'app', 'authSplashReadiness' => 'core'])
    @endif
    @include('partials.i18n-bootstrap')
    <meta name="robots" content="noindex, nofollow">
    <meta name="portal-scope" content="{{ \App\Support\PortalContext::current() ?? 'import' }}">
    @auth
        <meta name="user-id" content="{{ auth()->id() }}">
    @endauth
    @auth
        @php
            $preferenceFrontendPayload['densityPreview'] = $densityPreview ?? null;
        @endphp
        <script>
            (() => {
                const preferences = @js($preferenceFrontendPayload);
                const densityKeys = preferences.densityKeys || [];
                const initialDensity = preferences.densityPreview ?? null;
                const root = document.documentElement;
                const media = window.matchMedia('(prefers-color-scheme: dark)');
                const storageKey = 'adasi.sidebar.' + preferences.accountId;
                const DEFAULT_SIDEBAR_WIDTH = 256;
                const MIN_EXPANDED_SIDEBAR_WIDTH = 81;
                const MAX_STORED_SIDEBAR_WIDTH = 4096;
                const clampSidebarWidth = (value) => {
                    if (typeof value !== 'number' || !Number.isFinite(value)) return null;
                    const viewportCap = typeof window.innerWidth === 'number' && window.innerWidth > 0
                        ? Math.floor(window.innerWidth)
                        : MAX_STORED_SIDEBAR_WIDTH;
                    const maxAllowed = Math.max(MIN_EXPANDED_SIDEBAR_WIDTH, Math.min(MAX_STORED_SIDEBAR_WIDTH, viewportCap));
                    return Math.min(maxAllowed, Math.max(MIN_EXPANDED_SIDEBAR_WIDTH, Math.round(value)));
                };
                const applySidebarWidth = (width) => {
                    if (root.dataset.workspaceEmbed === 'true') {
                        root.style?.removeProperty?.('--sidebar-width');
                        delete root.dataset.sidebarNarrow;
                        return;
                    }
                    if (typeof width === 'number' && Number.isFinite(width) && width !== DEFAULT_SIDEBAR_WIDTH) {
                        root.style?.setProperty?.('--sidebar-width', `${width}px`);
                    } else {
                        root.style?.removeProperty?.('--sidebar-width');
                    }
                    if (typeof width === 'number' && width < 180) {
                        root.dataset.sidebarNarrow = 'true';
                    } else {
                        delete root.dataset.sidebarNarrow;
                    }
                };
                let sidebarCollapsed = preferences.sidebarState === 'collapsed';
                let sidebarWidth = null;
                let previewTheme = null;
                let previewDensity = densityKeys.includes(initialDensity) ? initialDensity : null;
                let previewAccent = null;
                let previewShellStyle = null;

                const writeSidebarCache = () => {
                    const nextPayload = { revision: preferences.sidebarRevision, collapsed: sidebarCollapsed };
                    if (sidebarWidth !== null) {
                        nextPayload.width = sidebarWidth;
                    }
                    window.localStorage.setItem(storageKey, JSON.stringify(nextPayload));
                };

                try {
                    const cached = JSON.parse(window.localStorage.getItem(storageKey) || 'null');
                    if (cached && typeof cached === 'object') {
                        if (cached.revision === preferences.sidebarRevision && typeof cached.collapsed === 'boolean') {
                            sidebarCollapsed = cached.collapsed;
                        }
                        sidebarWidth = clampSidebarWidth(cached.width);
                    }
                    writeSidebarCache();
                } catch (error) {
                    // Restricted storage falls back to the account preference for this page load.
                }

                applySidebarWidth(sidebarWidth);

                const THEME_KEYS = ['light', 'dark', 'system'];
                let savedTheme = preferences.theme;
                let preferenceRevision = Number.isFinite(Number(preferences.revision)) ? Number(preferences.revision) : 0;
                const savedDensity = densityKeys.includes(preferences.density) ? preferences.density : 'comfortable';
                const savedAccent = preferences.accent || 'brand';
                const accentKeys = preferences.accentKeys || ['brand'];
                const shellStyleKeys = preferences.shellStyleKeys || ['classic', 'slate'];
                const savedShellStyle = shellStyleKeys.includes(preferences.shellStyle) ? preferences.shellStyle : 'classic';
                const applyAccent = () => {
                    root.dataset.accent = previewAccent ?? savedAccent;
                    window.dispatchEvent(new CustomEvent('adasi:accent-change', { detail: { accent: root.dataset.accent } }));
                };
                const applyShellStyle = () => {
                    root.dataset.shell = previewShellStyle ?? savedShellStyle;
                    window.dispatchEvent(new CustomEvent('adasi:shell-change', { detail: { shellStyle: root.dataset.shell } }));
                };
                const applyTheme = () => {
                    const choice = previewTheme ?? savedTheme;
                    const effective = choice === 'system' ? (media.matches ? 'dark' : 'light') : choice;
                    root.dataset.theme = effective;
                    const csMeta = document.querySelector?.('meta[name="color-scheme"]');
                    if (csMeta) csMeta.setAttribute('content', effective);
                    window.dispatchEvent(new CustomEvent('adasi:theme-change', {
                        detail: { theme: effective, choice, preview: previewTheme !== null },
                    }));
                };
                const applyDensity = () => {
                    root.dataset.density = previewDensity ?? savedDensity;
                    window.dispatchEvent(new CustomEvent('adasi:density-change', { detail: { density: root.dataset.density } }));
                };

                root.dataset.sidebarCollapsed = String(window.matchMedia('(min-width: 992px)').matches && sidebarCollapsed);
                try {
                    const savedRail = window.localStorage['adasi.right_rail.' + preferences.accountId];
                    root.dataset.rightRailCollapsed = savedRail === 'collapsed' ? 'true' : 'false';
                } catch (error) {
                    root.dataset.rightRailCollapsed = 'false';
                }
                const quickFlowEnabled = Boolean(preferences.quickFlow);
                root.dataset.quickFlow = String(quickFlowEnabled);
                try { window.localStorage.setItem('adasi.quick_flow.' + preferences.accountId, String(quickFlowEnabled)); } catch (error) { /* Keep the in-memory state. */ }
                window.__adasiSidebarInitialCollapsed = sidebarCollapsed;
                window.AdasiSidebarPreferences = Object.freeze({
                    read: () => sidebarCollapsed,
                    write: (collapsed) => {
                        sidebarCollapsed = Boolean(collapsed);
                        try { writeSidebarCache(); } catch (error) { /* Keep the in-memory state. */ }
                    },
                    readWidth: () => sidebarWidth,
                    writeWidth: (width) => {
                        sidebarWidth = (width === null || width === undefined) ? null : clampSidebarWidth(Number(width));
                        applySidebarWidth(sidebarWidth);
                        try { writeSidebarCache(); } catch (error) { /* Keep the in-memory state. */ }
                    },
                    bounds: Object.freeze({
                        defaultWidth: DEFAULT_SIDEBAR_WIDTH,
                        minWidth: MIN_EXPANDED_SIDEBAR_WIDTH,
                        maxWidth: MAX_STORED_SIDEBAR_WIDTH,
                    }),
                });
                // Regional display is explicit and in-memory; raw values remain business inputs.
                const regional = Object.freeze({ ...(preferences.regional || {}) });
                const regionalRegistry = preferences.regionalRegistry || {};
                const displayZone = (() => {
                    const zone = regional.timezone;
                    if (typeof zone !== 'string' || zone === '' || zone === 'system') return 'system';
                    try {
                        new Intl.DateTimeFormat('en-GB', { timeZone: zone });
                        return zone;
                    } catch (error) {
                        return 'system';
                    }
                })();
                const displayMonthName = (month) => {
                    const displayLocale = root.lang === 'id' ? 'id-ID' : 'en-GB';
                    if (root.lang !== 'id' && typeof regionalRegistry.months?.[month - 1] === 'string') {
                        return regionalRegistry.months[month - 1];
                    }
                    return new Intl.DateTimeFormat(displayLocale, {
                        month: 'short',
                        timeZone: 'UTC',
                    }).format(new Date(Date.UTC(2000, month - 1, 1)));
                };
                const displayNumber = (text, profile = 'international') => {
                    const target = regional.number_format;
                    if (typeof text !== 'string' || !['international', 'indonesian'].includes(target)) return text;
                    const source = regionalRegistry.number_profiles?.[profile];
                    const destination = regionalRegistry.number_profiles?.[target];
                    if (!source || !destination) return text;
                    const parts = text.match(/^(\s*)([+-]?)([\d.,]+)(\s*)$/);
                    if (!parts) return text;
                    const decimalParts = parts[3].split(source.decimal);
                    if (decimalParts.length > 2 || (decimalParts.length === 2 && !/^\d+$/.test(decimalParts[1]))) return text;
                    const integer = decimalParts[0];
                    const groups = source.group ? integer.split(source.group) : [integer];
                    if (groups.length > 1 && (!/^\d{1,3}$/.test(groups[0]) || groups.slice(1).some(group => !/^\d{3}$/.test(group)))) return text;
                    if (groups.some(group => !/^\d+$/.test(group))) return text;
                    const digits = groups.join('');
                    const grouped = destination.group ? digits.replace(/\B(?=(\d{3})+(?!\d))/g, destination.group) : digits;
                    const fraction = decimalParts.length === 2 ? destination.decimal + decimalParts[1] : '';
                    return parts[1] + parts[2] + grouped + fraction + parts[4];
                };
                const displayDate = (value, profile = 'iso') => {
                    if (typeof value !== 'string') return value;
                    const parts = value.match(/^(\d{4})-(\d{2})-(\d{2})$/);
                    if (!parts) return value;
                    const year = Number(parts[1]), month = Number(parts[2]), day = Number(parts[3]);
                    const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
                    const days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
                    if (year < 1 || month < 1 || month > 12 || day < 1 || day > days[month - 1]) return value;
                    const choice = regional.date_format === 'system' || !regionalRegistry.date_formats?.includes(regional.date_format) ? profile : regional.date_format;
                    if (choice === 'human') return parts[3] + ' ' + displayMonthName(month) + ' ' + parts[1];
                    if (choice === 'dmy') return parts[3] + '/' + parts[2] + '/' + parts[1];
                    return value;
                };

                const displayTimestamp = (value, legacyRenderer) => {
                    if (typeof value !== 'string') return '-';
                    const match = value.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(Z|([+-])(\d{2}):(\d{2}))$/);
                    if (!match) return '-';

                    const source = {
                        year: Number(match[1]), month: Number(match[2]), day: Number(match[3]),
                        hour: Number(match[4]), minute: Number(match[5]), second: Number(match[6]),
                    };
                    const leap = source.year % 4 === 0 && (source.year % 100 !== 0 || source.year % 400 === 0);
                    const monthDays = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
                    if (source.year < 1 || source.month < 1 || source.month > 12 || source.day < 1 || source.day > monthDays[source.month - 1]
                        || source.hour > 23 || source.minute > 59 || source.second > 59
                        || (match[8] && (Number(match[9]) > 23 || Number(match[10]) > 59))
                        || !Number.isFinite(Date.parse(value))) return '-';

                    // Server-resolved zone: the global choice, or the Supplier Import work-location zone (any IANA id).
                    const timezone = displayZone;
                    const dateFormat = regionalRegistry.date_formats?.includes(regional.date_format) ? regional.date_format : 'system';
                    const timeFormat = ['system', '24h', '12h'].includes(regional.time_format) ? regional.time_format : 'system';
                    const explicitTimestampPreference = timezone !== 'system' || dateFormat !== 'system' || timeFormat !== 'system';

                    if (!explicitTimestampPreference) {
                        try {
                            return typeof legacyRenderer === 'function' ? String(legacyRenderer(value) ?? '-') : '-';
                        } catch (error) {
                            return '-';
                        }
                    }

                    let parts = source;
                    let suffix = '';
                    if (timezone !== 'system') {
                        try {
                            const instant = new Date(value);
                            const formatted = new Intl.DateTimeFormat('en-GB', {
                                timeZone: timezone, calendar: 'gregory', numberingSystem: 'latn',
                                year: 'numeric', month: '2-digit', day: '2-digit',
                                hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
                            }).formatToParts(instant);
                            const values = Object.fromEntries(formatted.map(part => [part.type, part.value]));
                            parts = {
                                year: Number(values.year), month: Number(values.month), day: Number(values.day),
                                hour: Number(values.hour) % 24, minute: Number(values.minute),
                            };
                            // Mirrors regional-sample.js zoneSuffix(): WIB for Jakarta, otherwise the offset at this instant.
                            if (timezone === 'Asia/Jakarta') {
                                suffix = 'WIB';
                            } else {
                                const wall = Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute, Number(values.second));
                                const offset = Math.round((wall - Math.floor(instant.getTime() / 1000) * 1000) / 60000);
                                const absolute = Math.abs(offset);
                                suffix = 'UTC' + (offset < 0 ? '-' : '+') + String(Math.floor(absolute / 60)).padStart(2, '0') + ':' + String(absolute % 60).padStart(2, '0');
                            }
                        } catch (error) {
                            return '-';
                        }
                    }

                    const year = String(parts.year).padStart(4, '0');
                    const month = String(parts.month).padStart(2, '0');
                    const day = String(parts.day).padStart(2, '0');
                    let dateText;
                    if (dateFormat === 'iso') dateText = year + '-' + month + '-' + day;
                    else if (dateFormat === 'dmy') dateText = day + '/' + month + '/' + year;
                    else {
                        const monthName = displayMonthName(parts.month);
                        dateText = day + ' ' + monthName + ' ' + year;
                    }

                    let timeText;
                    if (timeFormat === '12h') {
                        const hour = parts.hour % 12 || 12;
                        timeText = hour + ':' + String(parts.minute).padStart(2, '0') + (parts.hour < 12 ? ' AM' : ' PM');
                    } else {
                        timeText = String(parts.hour).padStart(2, '0') + ':' + String(parts.minute).padStart(2, '0');
                    }

                    return dateText + ' ' + timeText + (suffix ? ' ' + suffix : '');
                };

                window.AdasiPreferences = Object.freeze({
                    regional,
                    displayNumber,
                    displayDate,
                    displayTimestamp,
                    pageSize: Number(preferences.pageSize),
                    get theme() { return savedTheme; },
                    get revision() { return preferenceRevision; },
                    density: savedDensity,
                    accent: savedAccent,
                    shellStyle: savedShellStyle,
                    previewAccent: (value) => { if (accentKeys.includes(value)) { previewAccent = value; applyAccent(); } },
                    previewShellStyle: (value) => { if (shellStyleKeys.includes(value)) { previewShellStyle = value; applyShellStyle(); } },
                    previewTheme: (value) => { if (!THEME_KEYS.includes(value)) return; previewTheme = value; applyTheme(); },
                    commitTheme: (value, options = {}) => {
                        if (!THEME_KEYS.includes(value)) return;
                        savedTheme = value;
                        const nextRevision = Number(options?.revision);
                        if (Number.isFinite(nextRevision) && nextRevision > preferenceRevision) {
                            preferenceRevision = nextRevision;
                        }
                        const shouldPreserve = options?.preservePreview === true && previewTheme !== null;
                        if (!shouldPreserve) {
                            previewTheme = null;
                            applyTheme();
                        }
                        window.dispatchEvent(new CustomEvent('adasi:theme-committed', {
                            detail: { theme: savedTheme, explicit: options?.explicit === true, revision: preferenceRevision },
                        }));
                    },
                    previewDensity: (value) => { if (densityKeys.includes(value)) { previewDensity = value; applyDensity(); } },
                    restoreSaved: () => { previewTheme = null; previewDensity = null; previewAccent = null; previewShellStyle = null; applyTheme(); applyDensity(); applyAccent(); applyShellStyle(); },
                });
                applyTheme();
                applyDensity();
                applyAccent();
                applyShellStyle();
                media.addEventListener('change', () => { if ((previewTheme ?? savedTheme) === 'system') applyTheme(); });
            })();
        </script>
    @endauth
    <title>{{ ($isWorkspaceEmbed ?? false) ? (\App\Support\Ui\PageTitle::name($__env->yieldContent('title', '')) ?: \App\Support\Ui\PageTitle::PRODUCT) : \App\Support\Ui\PageTitle::document($__env->yieldContent('title', '')) }}</title>

    {{-- Favicon --}}
    <link rel="icon" href="{{ asset('assets/images/logo-adasi.png') }}" type="image/png">
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>

    {{-- ADASI Alert Theme --}}
    <link rel="stylesheet" href="{{ asset('assets/css/adasi-alert.css') }}?v={{ filemtime(public_path('assets/css/adasi-alert.css')) }}">


    {{-- Tailwind design foundation + Alpine entry --}}
    @include('partials.loader-logo')
    @stack('early-modules')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('styles')
    @if(($isWorkspaceShell ?? false) || ($isWorkspaceEmbed ?? false) || \App\Support\WorkspaceShell::enabled())
        <style>
            @view-transition {
                navigation: none;
            }
        </style>
    @endif
</head>

<body
    x-data="adasiShell"
    x-on:ui-sidebar-toggle.window="handleSidebarToggleEvent($event)"
    x-on:ui-sidebar-close.window="closeMobileSidebarNoFocus"
    x-on:ui-sidebar-locate.window="handleSidebarLocateEvent($event)"
    x-on:keydown.escape.window="closeMobileSidebarDefault"
    x-effect="syncBodyNavOpen"
>
    @if(!($isWorkspaceEmbed ?? false))
        <x-ui.auth-splash :error="isset($exception)" />
    @endif
    <a href="#main-content" class="ui-skip-link">{{ __('navigation.skip') }}</a>
    @php
        $initNotifCount = 0;
        $initChatCount = 0;
        $dashboardUrl = url('/');
        if (auth()->check()) {
            $roleDashboardRoute = auth()->user()->role
                ? auth()->user()->role . '.dashboard'
                : 'dashboard';
            $dashboardUrl = \App\Support\PortalContext::dashboard(auth()->user(), absolute: true);
        }
    @endphp
    @if(!($isWorkspaceEmbed ?? false))
        {{-- Sidebar --}}
        @include('partials.sidebar')

        {{-- Mobile Overlay --}}
        <div
            class="sidebar-overlay"
            id="sidebarOverlay"
            x-bind:class="mobileOverlayClass"
            x-on:click="closeMobileSidebar()"
            aria-hidden="true"
        ></div>
    @endif

    {{-- Main Wrapper --}}
    @php
        $shellChromeActive = !($isWorkspaceEmbed ?? false) && \App\Support\Ui\ShellChrome::enabled() && is_array($shellChromePayload ?? null);
    @endphp
    <div class="main-wrapper" id="mainWrapper" x-bind:class="mainWrapperClass">
        @if(!($isWorkspaceEmbed ?? false))
            {{-- Navbar --}}
            @include('partials.navbar')
            @auth
                <x-ui.session-expired-modal />
            @endauth
        @endif

        @if($isWorkspaceShell ?? false)
            @if($shellChromeActive)
                <div class="shell-workspace-body" data-shell-workspace-body>
                    <div class="shell-workspace-main" data-shell-workspace-main>
                        @include('partials.workspace-session-bar')

                        {{-- Workspace Iframe Stage --}}
                        <main class="content-area workspace-stage" id="main-content" data-workspace-stage tabindex="-1">
                            @yield('content')
                        </main>
                    </div>
                    @include('partials.shell-right-rail')
                </div>
            @else
                @include('partials.workspace-session-bar')

                {{-- Workspace Iframe Stage --}}
                <main class="content-area workspace-stage" id="main-content" data-workspace-stage tabindex="-1">
                    @yield('content')
                </main>
            @endif
        @else
            @if($shellChromeActive)
                <div class="shell-workspace-body" data-shell-workspace-body>
                    {{-- Content Area --}}
                    <main class="content-area ui-page-fade" id="main-content" tabindex="-1">
                        <div class="content-container">
                            @include('partials.alerts')
                            @yield('content')
                        </div>
                    </main>
                    @include('partials.shell-right-rail')
                </div>
            @else
                {{-- Content Area --}}
                <main class="content-area ui-page-fade" id="main-content" tabindex="-1">
                    <div class="content-container">
                        @include('partials.alerts')
                        @yield('content')
                    </div>
                </main>
            @endif
        @endif

        @if($shellChromeActive)
            @include('partials.shell-status-bar')
        @endif
    </div>

    @if(!($isWorkspaceEmbed ?? false))
        @include('partials.chat-drawer')
        <x-ui.smart-panel />
        @if($shellChromeActive)
            @include('partials.shell-utility-drawer')
        @endif
        <x-ui.toast-container context="app" />
        <x-ui.image-lightbox />
        <x-ui.pdf-viewer-modal />
    @endif

    <script>
        window.initAdasiTooltips = function (root = document) {
            window.AdasiTooltip?.refresh?.(root);
        };

        document.addEventListener('DOMContentLoaded', () => window.initAdasiTooltips());

        document.addEventListener('animationend', (event) => {
            if (event.animationName === 'ui-page-fade-in' && event.target instanceof Element) {
                event.target.classList.remove('ui-page-fade');
            }
        });

        // Drop any active page-fade animation before a dialog opens so no ancestor stalls mid-transition.
        document.addEventListener('adasi:modal-show', (event) => {
            if (!(event.target instanceof Element)) {
                return;
            }
            let ancestor = event.target.parentElement;
            while (ancestor) {
                if (ancestor.classList?.contains('ui-page-fade')) {
                    ancestor.classList.remove('ui-page-fade');
                }
                ancestor = ancestor.parentElement;
            }
        });
    </script>

    {{-- ADASI Alert Runtime --}}
    <script src="{{ asset('assets/js/adasi-alert.js') }}?v={{ filemtime(public_path('assets/js/adasi-alert.js')) }}" defer></script>

    @unless(app()->isProduction() || config('app.env') === 'production')
    {{-- Ngrok browser warning bypass for internal async requests --}}
    <script>
        (() => {
            const headerName = 'ngrok-skip-browser-warning';
            const headerValue = 'true';

            const isInternalUrl = (url) => {
                try {
                    return new URL(url, window.location.href).origin === window.location.origin;
                } catch (error) {
                    return false;
                }
            };

            const mergeHeaders = (...headerSets) => {
                const headers = new Headers();

                headerSets
                    .filter(Boolean)
                    .forEach((headerSet) => {
                        new Headers(headerSet).forEach((value, key) => {
                            headers.set(key, value);
                        });
                    });

                if (!headers.has(headerName)) {
                    headers.set(headerName, headerValue);
                }

                return headers;
            };

            if (window.fetch) {
                const originalFetch = window.fetch.bind(window);

                window.fetch = (input, init = {}) => {
                    const targetUrl = input instanceof Request ? input.url : input;

                    if (!isInternalUrl(targetUrl)) {
                        return originalFetch(input, init);
                    }

                    return originalFetch(input, {
                        ...init,
                        headers: mergeHeaders(input instanceof Request ? input.headers : null, init.headers),
                    });
                };
            }
        })();
    </script>
    @endunless

    {{-- Custom JS --}}
    @if(!($isWorkspaceEmbed ?? false))
    <script>
        @auth
            let badgeFetchActive = false;
            let lastBadgeFetchAt = 0;
            const BADGE_VISIBILITY_THROTTLE_MS = 5000;

            function isPusherConnected() {
                return window.Echo?.connector?.pusher?.connection?.state === 'connected';
            }

            function updateBadges() {
                if (badgeFetchActive || document.hidden === true || (document.visibilityState && document.visibilityState === 'hidden') || window.AdasiSessionSync?.isSessionExpired?.()) {
                    return;
                }

                badgeFetchActive = true;
                lastBadgeFetchAt = Date.now();
                const headers = {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Adasi-Session-Check': 'passive',
                };

                // Notification badge
                const notifSignal = typeof AbortSignal?.timeout === 'function' ? AbortSignal.timeout(8000) : undefined;
                const notifPromise = fetch("{{ route('notifications.unread-count') }}", {
                    headers,
                    priority: 'low',
                    ...(notifSignal ? { signal: notifSignal } : {}),
                })
                    .then(r => {
                        window.AdasiSessionSync?.handlePollResponse(r);
                        return r.ok ? r.json() : null;
                    })
                    .then(data => {
                        if (!data) return;
                        document.querySelectorAll('.notif-badge').forEach(badge => {
                            const label = data.count > 0
                                ? window.AdasiI18n.choice('js.notification.unread_count', Number(data.count), { count: data.count })
                                : window.AdasiI18n.t('js.notification.button_label');
                            if (data.count > 0) {
                                badge.textContent = data.count;
                                badge.classList.remove('tw:hidden');
                            } else {
                                badge.classList.add('tw:hidden');
                            }
                            badge.closest('button[data-ui-dropdown-trigger]')?.setAttribute('aria-label', label);
                        });

                        if (typeof updateNotificationCategoryBadges === 'function') {
                            updateNotificationCategoryBadges(data.category_counts);
                        }

                        if (typeof window.syncNotificationPollingState === 'function') {
                            window.syncNotificationPollingState(data);
                        }
                    })
                    .catch(() => {});

                // Chat badge
                @if(auth()->user()->isPurchasing() || \App\Support\PortalContext::isImport(auth()->user()))
                    const chatSignal = typeof AbortSignal?.timeout === 'function' ? AbortSignal.timeout(8000) : undefined;
                    const chatPromise = fetch("{{ route('conversations.unread-count') }}", {
                        headers,
                        priority: 'low',
                        ...(chatSignal ? { signal: chatSignal } : {}),
                    })
                        .then(r => {
                            window.AdasiSessionSync?.handlePollResponse(r);
                            return r.ok ? r.json() : null;
                        })
                        .then(data => {
                            if (!data) return;
                            document.querySelectorAll('.chat-badge').forEach(badge => {
                                badge.setAttribute('aria-label', window.AdasiI18n.t('js.shell.unread_chats', { count: data.count }));
                                const sidebarLink = badge.closest('.sidebar-link');
                                if (sidebarLink) {
                                    sidebarLink.setAttribute(
                                        'aria-label',
                                        window.AdasiI18n.choice('js.shell.chat_link', Number(data.count), { count: data.count })
                                    );
                                }
                                if (data.count > 0) {
                                    badge.textContent = data.count;
                                    badge.classList.remove('tw:hidden');
                                } else {
                                    badge.classList.add('tw:hidden');
                                }
                            });
                        })
                        .catch(() => {});

                    Promise.allSettled([notifPromise, chatPromise]).finally(() => {
                        badgeFetchActive = false;
                    });
                @else
                    notifPromise.finally(() => {
                        badgeFetchActive = false;
                    });
                @endif
            }

            // Run after initial page assets have completely finished loading to avoid holding tab spinner
            if (document.readyState === 'complete') {
                setTimeout(updateBadges, 1000);
            } else {
                window.addEventListener('load', () => {
                    setTimeout(updateBadges, 1000);
                });
            }

            // Adaptive polling: skip hidden tabs and 30s ticks while Pusher WebSocket is connected (reconcile every 300s as fallback)
            let pollTicksSinceSync = 0;
            setInterval(() => {
                if (document.hidden === true) {
                    return;
                }
                pollTicksSinceSync += 1;
                if (isPusherConnected() && pollTicksSinceSync < 10) {
                    return;
                }
                pollTicksSinceSync = 0;
                updateBadges();
            }, 30000);

            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState !== 'visible' || document.hidden === true) {
                    return;
                }
                if (isPusherConnected()) {
                    return;
                }
                if (Date.now() - lastBadgeFetchAt < BADGE_VISIBILITY_THROTTLE_MS) {
                    return;
                }
                pollTicksSinceSync = 0;
                updateBadges();
            });

            window.addEventListener('adasi:session-restored', () => {
                pollTicksSinceSync = 0;
                lastBadgeFetchAt = 0;
                updateBadges();
            });
        @endauth
    </script>
    @endif
    @auth
        @if(auth()->user()->role === 'purchasing')
            <script>
                document.addEventListener('click', (event) => {
                    const link = event.target.closest('a[href]');

                    if (!link || event.defaultPrevented || event.button !== 0) {
                        return;
                    }

                    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                        return;
                    }

                    if (
                        link.target && link.target !== '_self'
                        || link.hasAttribute('download')
                        || link.closest('.sidebar-menu')
                        || link.hasAttribute('data-chat-drawer')
                        || link.hasAttribute('data-open-chat-conversation')
                        || link.hasAttribute('data-ui-dropdown-trigger')
                        || link.hasAttribute('data-ui-tab')
                        || link.hasAttribute('popovertarget')
                        || link.hasAttribute('data-ui-modal-open')
                        || link.hasAttribute('data-ui-modal-close')
                    ) {
                        return;
                    }

                    // A projected link hides its path and query in favoriteContext; add return_url to the internal URL.
                    const rawHref = link.getAttribute('href');
                    const href = window.AdasiPortalLinks?.toInternal?.(rawHref) || rawHref;

                    if (!href || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('mailto:') || href.startsWith('tel:')) {
                        return;
                    }

                    const targetUrl = new URL(href, window.location.origin);
                    const listPaths = new Set(@json(\App\Support\PurchasingNavigation::listRoutePaths()));

                    if (
                        targetUrl.origin !== window.location.origin
                        || !targetUrl.pathname.startsWith(@js(\App\Support\PortalPath::httpPath(\App\Support\PortalPath::path('purchasing/'))))
                        || targetUrl.pathname.startsWith(@js(\App\Support\PortalPath::httpPath(\App\Support\PortalPath::path('purchasing/export/'))))
                        || listPaths.has(targetUrl.pathname)
                        || targetUrl.searchParams.has('return_url')
                    ) {
                        return;
                    }

                    const currentUrl = new URL(window.location.href);
                    currentUrl.searchParams.delete('return_url');
                    currentUrl.searchParams.delete('_embed');
                    targetUrl.searchParams.set('return_url', currentUrl.toString());
                    link.href = targetUrl.toString();
                }, true);
            </script>
        @endif
    @endauth
    {{-- Global: Pencegahan Double Submit & Single-Button Spinner --}}
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            document.addEventListener('submit', function (e) {
                const form = e.target;
                if (!(form instanceof HTMLFormElement)) return;

                // AJAX forms manage their own loading state and duplicate-submit guard.
                if (form.hasAttribute('data-managed-submit')) return;

                // Confirmation and client-validation handlers that preventDefault() must not lock the form
                // unless async-form-submit explicitly took over submission via data-async-submitting.
                if (e.defaultPrevented && form.dataset.asyncSubmitting !== 'true') return;

                // Skip forms already marked as submitting.
                if (form.dataset.submitting === 'true') {
                    e.preventDefault();
                    return;
                }

                form.dataset.submitting = 'true';

                // Disabled submit controls are omitted from the request payload.
                // Preserve the clicked button's name/value before disabling all
                // submit buttons so named actions (for example generate_pos or
                // submit) still reach the server.
                const submitter = e.submitter;
                let submitterMirror = null;
                if (submitter && submitter.name) {
                    const previousMirror = form.querySelector('[data-submit-submitter-mirror]');
                    if (previousMirror) previousMirror.remove();

                    submitterMirror = document.createElement('input');
                    submitterMirror.type = 'hidden';
                    submitterMirror.name = submitter.name;
                    submitterMirror.value = submitter.value;
                    submitterMirror.setAttribute('data-submit-submitter-mirror', 'true');
                    form.appendChild(submitterMirror);
                }

                // Apply loading state ONLY to the clicked submitter button.
                const activeSubmitter = submitter || form._lastClickedButton;
                if (activeSubmitter && !activeSubmitter.hasAttribute('data-no-auto-spinner')) {
                    if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
                        window.AdasiButton.startLoading(activeSubmitter);
                    } else if (activeSubmitter.tagName === 'BUTTON') {
                        activeSubmitter.dataset.originalHtml = activeSubmitter.innerHTML;
                        const icon = activeSubmitter.querySelector('.ui-icon');
                        const closestSpan = icon ? icon.closest('span') : null;
                        const iconTarget = (closestSpan && closestSpan !== activeSubmitter && closestSpan.textContent.trim() === '' && !closestSpan.querySelector(':scope > span'))
                            ? closestSpan
                            : icon;
                        const spinner = document.createElement('span');
                        spinner.className = 'ui-spinner';
                        spinner.setAttribute('aria-hidden', 'true');
                        if (iconTarget && iconTarget.parentNode) {
                            iconTarget.style.display = 'none';
                            iconTarget.parentNode.insertBefore(spinner, iconTarget);
                        } else {
                            spinner.classList.add('tw:mr-1.5');
                            activeSubmitter.prepend(spinner);
                        }
                    }
                }

                // Disable all submit buttons inside the form. Sibling buttons retain their original markup.
                if (window.AdasiButton && typeof window.AdasiButton.disableSiblingButtons === 'function') {
                    window.AdasiButton.disableSiblingButtons(form, activeSubmitter);
                }
                const buttons = form.querySelectorAll('button[type="submit"], input[type="submit"]');
                buttons.forEach(function (btn) {
                    btn.disabled = true;
                });

                // Safety reset after 60 seconds if the request fails or times out.
                const safetyTimeoutMs = (window.AdasiButton && window.AdasiButton.TIMEOUT_MS) ? window.AdasiButton.TIMEOUT_MS : 60000;
                if (form._submitGuardTimeout) {
                    clearTimeout(form._submitGuardTimeout);
                }
                form._submitGuardTimeout = setTimeout(function () {
                    delete form._submitGuardTimeout;
                    form.dataset.submitting = 'false';
                    if (window.AdasiButton && typeof window.AdasiButton.resetForm === 'function') {
                        window.AdasiButton.resetForm(form);
                    } else {
                        buttons.forEach(function (btn) {
                            btn.disabled = false;
                            if (btn.tagName === 'BUTTON' && btn.dataset.originalHtml) {
                                btn.innerHTML = btn.dataset.originalHtml;
                                delete btn.dataset.originalHtml;
                            }
                        });
                    }
                    if (submitterMirror) submitterMirror.remove();
                }, safetyTimeoutMs);
            });
        });
    </script>

    {{-- Async export: server-side generation, automatic download, no page refresh. --}}
    <script src="{{ asset('assets/js/async-export.js') }}?v={{ file_exists(public_path('assets/js/async-export.js')) ? filemtime(public_path('assets/js/async-export.js')) : '1' }}" defer></script>

    {{-- Shared Excel export preview script. --}}
    <script>
        document.addEventListener('click', function (e) {
            const exportBtn = e.target.closest('a[href*="/export/"][data-export-confirm]');
            if (!exportBtn || e.defaultPrevented || e.button !== 0) {
                return;
            }

            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
                return;
            }

            if (exportBtn.dataset.quickFlow === 'true' || window.AdasiQuickFlow?.isEnabled?.(exportBtn, 'export')) {
                return;
            }

            e.preventDefault();

            if (window.exportConfirmationOpen) {
                return;
            }

            window.exportConfirmationOpen = true;

            let recordsTotal = 'all';

            AdasiAlert.confirm({
                title: @js(__('navigation.excel_confirm')),
                text: @js(__('navigation.excel_help')),
                confirmText: @js(__('js.actions.yes_export')),
                cancelText: @js(__('common.actions.cancel'))
            }).then((result) => {
                window.exportConfirmationOpen = false;

                if (!result.isConfirmed) {
                    return;
                }

                window.location.href = exportBtn.href;
            }).catch(() => {
                window.exportConfirmationOpen = false;
            });
        });
    </script>

    {{-- Keyboard Shortcuts --}}
    <script>
        document.addEventListener('keydown', function (e) {
            if (e.defaultPrevented) {
                return;
            }
            const active = document.activeElement;
            if (active && (['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName) || active.isContentEditable)) {
                return;
            }
            if (document.querySelector('dialog[open], .modal.show')) {
                return;
            }

            if (e.altKey && (e.code === 'BracketLeft' || e.key === '[')) {
                const prevLink = document.querySelector('a[data-record-nav="prev"][href]');
                if (prevLink) {
                    e.preventDefault();
                    prevLink.click();
                }
                return;
            }

            if (e.altKey && (e.code === 'BracketRight' || e.key === ']')) {
                const nextLink = document.querySelector('a[data-record-nav="next"][href]');
                if (nextLink) {
                    e.preventDefault();
                    nextLink.click();
                }
                return;
            }

            // Alt + D -> Dashboard
            if (e.altKey && e.key.toLowerCase() === 'd') {
                e.preventDefault();
                const dashUrl = @json($dashboardUrl);
                let parentShell = null;
                if (document.documentElement.dataset.workspaceEmbed === 'true') {
                    try {
                        if (window.parent?.location?.origin === window.location.origin) {
                            parentShell = window.parent.AdasiWorkspaceShell || null;
                        }
                    } catch (err) {
                        parentShell = null;
                    }
                }
                if (window.AdasiWorkspaceShell) {
                    window.AdasiWorkspaceShell.openUrl(dashUrl);
                } else if (parentShell) {
                    parentShell.openUrl(dashUrl);
                } else {
                    window.location.href = dashUrl;
                }
            }

            // ? -> Modal Shortcut. A data grid registered later on this document opens its own, fuller
            // help and marks the event handled; this page-level help runs only when nothing claimed the key.
            if (e.key === '?') {
                setTimeout(function () {
                    if (e.defaultPrevented || document.querySelector('dialog[open], .modal.show')) {
                        return;
                    }
                    showGlobalShortcutHelp();
                }, 0);
            }
        });

        function showGlobalShortcutHelp() {
            AdasiAlert.info({
                title: @js(__('navigation.keyboard_shortcuts')),
                html: `
                    <div class="tw:text-start">
                        <table class="ui-table ui-table--borderless ui-table--sm tw:mb-0">
                            <thead>
                                <tr>
                                    <th scope="col" class="tw:w-2/5">{{ __('navigation.keyboard_shortcuts') }}</th>
                                    <th scope="col">{{ __('common.table.action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td><kbd>Alt + D</kbd></td>
                                    <td>{{ __('navigation.back_dashboard') }}</td>
                                </tr>
                                <tr>
                                    <td><kbd>Alt + [</kbd></td>
                                    <td>{{ __('navigation.shortcut_prev_record') }}</td>
                                </tr>
                                <tr>
                                    <td><kbd>Alt + ]</kbd></td>
                                    <td>{{ __('navigation.shortcut_next_record') }}</td>
                                </tr>
                                <tr>
                                    <td><kbd>?</kbd></td>
                                    <td>{{ __('navigation.open_help') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                `,
                confirmText: @js(__('common.actions.close'))
            });
        }
    </script>

    @php
    $realtimeTransportConfig = \App\Support\Negotiation\NegotiationFeatures::realtimeTransportConfig();
@endphp

@auth
    @if($realtimeTransportConfig !== null && !($isWorkspaceEmbed ?? false))
        {{-- Laravel Echo + Pusher Channels --}}
        <script src="https://cdn.jsdelivr.net/npm/pusher-js@8.4.0/dist/web/pusher.min.js" integrity="sha384-F0kpynobTwTZnUdhUu3W6P6QcdLW2hKKDTh6ECx+p/osH1JYIKlYqUjNc4ObdiTj" crossorigin="anonymous"></script>
        <script src="https://cdn.jsdelivr.net/npm/laravel-echo@1.19.0/dist/echo.iife.js" integrity="sha384-ScNZkQp2Eq+lxW1uQEWSn+2+fQYxKc1pCX6Vl1lxSRzJBvJ5DRR98jdTDqdde2iX" crossorigin="anonymous"></script>

        <script>
            (() => {
                const csrfToken =
                    document.querySelector('meta[name="csrf-token"]')?.content;

                const userId =
                    document.querySelector('meta[name="user-id"]')?.content;

                const readUrlBase =
                    @json(route('notifications.read', '__NOTIFICATION_ID__'));

                const allowedCategories = new Set(
                    @json(array_keys(\App\Support\NotificationCategory::options()))
                );

                if (!window.Echo || !window.Pusher || !csrfToken || !userId) {
                    return;
                }

                const readUrlFor = (id) => id
                    ? readUrlBase.replace(
                        '__NOTIFICATION_ID__',
                        encodeURIComponent(String(id))
                    )
                    : null;

                const navigateNotificationTarget = async (rawUrl) => {
                    if (!rawUrl) return { navigated: false, inShell: false };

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
                };

                const markReadAndRedirect = async (readUrl, notificationId = null) => {
                    if (!readUrl) return;

                    try {
                        const activeCsrfToken =
                            document.querySelector('meta[name="csrf-token"]')?.content || csrfToken;
                        const response = await fetch(readUrl, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': activeCsrfToken,
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                        });

                        window.AdasiSessionSync?.handlePollResponse?.(response);

                        const data = response.ok
                            ? await response.json()
                            : null;

                        if (!data) return;

                        if (typeof window.syncNotificationReadState === 'function') {
                            window.syncNotificationReadState(data, notificationId);
                        } else if (typeof updateBadges === 'function') {
                            updateBadges();
                        }

                        if (data.redirect) {
                            await navigateNotificationTarget(data.redirect);
                        }
                    } catch (error) {
                        // Polling remains the fallback delivery path.
                    }
                };

                const createNotificationItem = (
                    notification,
                    category,
                    readUrl,
                    showCategory = false
                ) => {
                    // Mirrors the server markup in partials/notification-panel.blade.php.
                    const item = document.createElement('li');

                    item.className = 'notification-item';
                    item.dataset.notificationItem = '';
                    item.dataset.notificationCategory = category;
                    item.dataset.notificationUnread = '1';
                    item.dataset.notificationId = String(notification.id);

                    const main = document.createElement('button');

                    main.type = 'button';
                    main.className = 'notification-item__main ui-focus-ring';
                    main.dataset.notificationReadUrl = readUrl;
                    main.dataset.notificationId = String(notification.id);

                    const categoryTab = document.querySelector(
                        `[data-notification-category="${CSS.escape(category)}"]`
                    );
                    const categoryIcon = categoryTab?.querySelector('.ui-icon');
                    const icon = categoryIcon?.cloneNode(true)
                        || document.querySelector('.notification-menu-heading .ui-icon')?.cloneNode(true);

                    if (icon) {
                        icon.classList.add('notification-item__icon');
                        icon.setAttribute('width', '20');
                        icon.setAttribute('height', '20');
                    }

                    const body = document.createElement('span');
                    body.className = 'notification-item__body';

                    const titleText = String(
                        notification.title ||
                        @js(__('common.notification.single'))
                    );

                    const title = document.createElement('span');
                    title.className = 'notification-item__title';

                    const dot = document.createElement('span');
                    dot.className = 'notification-item__dot';
                    dot.setAttribute('aria-hidden', 'true');
                    dot.dataset.notificationNewBadge = '';

                    const newLabel = document.createElement('span');
                    newLabel.className = 'tw:sr-only';
                    newLabel.dataset.notificationNewBadge = '';
                    newLabel.textContent = @js(__('common.states.new').':');

                    title.append(dot, newLabel, document.createTextNode(titleText));

                    const message = document.createElement('span');
                    message.className = 'notification-item__message';
                    message.textContent = String(notification.message || '-');

                    const meta = document.createElement('span');
                    meta.className = 'notification-item__meta';

                    if (showCategory) {
                        const categoryLabel = (categoryTab?.dataset.notificationCategoryTitle || categoryTab?.querySelector('.notification-tab__label')?.textContent || '').trim();
                        if (categoryLabel) {
                            const catChip = document.createElement('span');
                            catChip.className = 'tw:inline-flex tw:items-center tw:gap-1';
                            const metaIcon = categoryIcon?.cloneNode(true);
                            if (metaIcon) {
                                catChip.append(metaIcon);
                            }
                            catChip.append(document.createTextNode(categoryLabel));
                            const separator = document.createElement('span');
                            separator.setAttribute('aria-hidden', 'true');
                            separator.textContent = '\u00B7';
                            meta.append(catChip, separator);
                        }
                    }

                    const time = document.createElement('time');
                    time.dateTime = new Date().toISOString();
                    time.textContent = @js(__('navigation.just_now'));
                    meta.append(time);

                    body.append(title, message, meta);

                    if (icon) main.append(icon);
                    main.append(body);

                    const markLabel = @js(__('common.notification.mark_one'));
                    const mark = document.createElement('button');

                    mark.type = 'button';
                    mark.className = 'notification-item__mark ui-focus-ring';
                    mark.dataset.notificationMarkOne = '';
                    mark.dataset.notificationMarkUrl = readUrl;
                    mark.setAttribute('aria-label', `${markLabel}: ${titleText}`);
                    mark.dataset.uiTooltip = markLabel;
                    mark.dataset.uiTooltipPlacement = 'left';
                    mark.innerHTML = @json(\App\View\Components\Ui\Icon::html(new \Illuminate\View\ComponentAttributeBag(['name' => 'check'])));

                    item.append(main, mark);

                    return item;
                };

                const ensureTodayList = (pane, paneCategory) => {
                    const existing = pane.querySelector(
                        '[data-notification-group="today"] .notification-group-list'
                    );

                    if (existing) {
                        return existing;
                    }

                    const headingId = `notif-group-${paneCategory}-today`;
                    const section = document.createElement('section');
                    section.className = 'notification-group';
                    section.dataset.notificationGroup = 'today';
                    section.setAttribute('aria-labelledby', headingId);

                    const heading = document.createElement('h3');
                    heading.className = 'notification-group-heading';
                    heading.id = headingId;
                    heading.textContent = @js(__('common.notification.group_today'));

                    const list = document.createElement('ul');
                    list.className = 'notification-group-list';
                    list.setAttribute('role', 'list');

                    section.append(heading, list);
                    pane.prepend(section);

                    if (!pane.querySelector('[data-notification-unread-empty]')) {
                        const unreadEmpty = document.createElement('div');
                        unreadEmpty.className = 'notification-unread-empty';
                        unreadEmpty.dataset.notificationUnreadEmpty = '';
                        unreadEmpty.innerHTML = @json(\App\View\Components\Ui\Icon::html(new \Illuminate\View\ComponentAttributeBag(['name' => 'check-check', 'size' => 'lg', 'class' => 'notification-empty-state__icon'])));
                        const unreadTitle = document.createElement('div');
                        unreadTitle.className = 'notification-empty-state__title';
                        unreadTitle.textContent = @js(__('common.notification.empty_unread'));
                        unreadEmpty.append(unreadTitle);
                        pane.append(unreadEmpty);
                    }

                    return list;
                };

                const insertNotification = (
                    notification,
                    readUrl
                ) => {
                    const summaryContainer = document.querySelector(
                        '[data-notification-summary-container]'
                    );

                    if (
                        summaryContainer?.dataset.notificationSummaryState
                        === 'loading'
                    ) {
                        summaryContainer.dataset.notificationSummaryDirty = 'true';
                    }

                    if (!document.querySelector('#notif-pane-all')) {
                        return;
                    }

                    const category =
                        allowedCategories.has(
                            notification.category
                        ) &&
                        notification.category !== 'all'
                            ? notification.category
                            : 'other';

                    ['all', category].forEach(
                        (paneCategory) => {
                            const pane =
                                document.querySelector(
                                    `#notif-pane-${paneCategory}`
                                );

                            if (
                                !pane ||
                                pane.querySelector(
                                    `[data-notification-id="${CSS.escape(
                                        String(notification.id)
                                    )}"]`
                                )
                            ) {
                                return;
                            }

                            pane
                                .querySelector(
                                    '[data-notification-empty]'
                                )
                                ?.remove();

                            ensureTodayList(pane, paneCategory).prepend(
                                createNotificationItem(
                                    notification,
                                    category,
                                    readUrl,
                                    paneCategory === 'all'
                                )
                            );
                        }
                    );

                    const dropdown = document.querySelector('[data-notification-dropdown]');
                    window.syncNotificationHeader?.(dropdown);
                    window.syncNotificationMarkButton?.(dropdown);
                    window.AdasiTooltip?.refresh?.(dropdown);
                };

                const isExportLifecycleNotification = (
                    notification
                ) => [
                    'export.completed',
                    'export.failed',
                ].includes(notification.event) &&
                    Boolean(notification.export_job_id);

                const shouldSuppressTransientNotification = (
                    notification
                ) => Boolean(
                    window.AdasiAsyncExport
                        ?.isTrackingNotification?.(notification)
                );

                const showTransientNotification = (
                    notification,
                    readUrl
                ) => {
                    if (shouldSuppressTransientNotification(notification)) {
                        return;
                    }

                    if (!window.AdasiToast) return;

                    const sourceEvent =
                        typeof notification.event === 'string'
                            ? notification.event
                            : '';
                    const silenceAction = sourceEvent
                        ? [{
                            label: @js(__('common.notification.dont_show_again')),
                            variant: 'secondary',
                            onClick: async () => {
                                try {
                                    const response = await fetch(
                                        @js(route('profile.notifications.silence')),
                                        {
                                            method: 'PATCH',
                                            credentials: 'same-origin',
                                            headers: {
                                                'Content-Type': 'application/json',
                                                Accept: 'application/json',
                                                'X-Requested-With': 'XMLHttpRequest',
                                                'X-CSRF-TOKEN': csrfToken,
                                            },
                                            body: JSON.stringify({ event: sourceEvent }),
                                        }
                                    );
                                    const payload = await response.json().catch(() => ({}));
                                    if (!response.ok || payload.success !== true) {
                                        throw new Error('silence_failed');
                                    }
                                    AdasiToast.show({ type: 'success', message: payload.message });
                                } catch {
                                    AdasiToast.show({
                                        type: 'error',
                                        message: @js(__('common.notification.silence_failed')),
                                    });
                                }
                            },
                        }]
                        : [];

                    AdasiToast.show({
                        type: 'message',
                        title:
                            notification.title ||
                            @js(__('common.notification.new')),
                        message:
                            notification.message ||
                            '',
                        timestamp: @js(__('navigation.just_now')),
                        icon:
                            notification.icon ||
                            'bell',
                        maxActions: silenceAction.length ? 3 : 2,
                        actions: [
                            ...silenceAction,
                            {
                                label: @js(__('common.notification.dismiss_action')),
                                variant: 'secondary',
                            },
                            {
                                label: @js(__('common.actions.view')),
                                variant: 'primary',
                                onClick: () =>
                                    markReadAndRedirect(
                                        readUrl,
                                        notification.id
                                    ),
                            },
                        ],
                    });
                };

                const deliverTransientNotification = (
                    notification,
                    readUrl
                ) => {
                    if (isExportLifecycleNotification(notification)) {
                        window.setTimeout(
                            () => showTransientNotification(
                                notification,
                                readUrl
                            ),
                            750
                        );
                        return;
                    }

                    showTransientNotification(notification, readUrl);
                };

                const transportConfig = @json($realtimeTransportConfig);
                const publishNegotiationSignalState = (connected, state = null) => {
                    const payload = {
                        connected: Boolean(connected),
                        state: typeof state === 'string' && state !== '' ? state : (connected ? 'connected' : 'disconnected'),
                    };
                    window.__adasiNegotiationSignalState = payload;
                    window.dispatchEvent(
                        new CustomEvent('adasi:negotiation-signal-state', {
                            detail: payload,
                        })
                    );
                    window.AdasiWorkspaceShell?.broadcastNegotiationSignalState?.(payload);
                };

                try {
                    const echoOptions = {
                        ...transportConfig,
                        enabledTransports: ['ws', 'wss'],
                        authEndpoint: @js(url('/broadcasting/auth')),
                        auth: {
                            headers: {
                                'X-CSRF-TOKEN': csrfToken
                            }
                        }
                    };

                    window.Echo = new Echo(echoOptions);

                    const userChannel = window.Echo.private(
                        'App.Models.User.' + userId
                    );

                    userChannel.notification(
                            (notification) => {
                                const readUrl =
                                    readUrlFor(
                                        notification.id
                                    );

                                if (!readUrl) return;

                                insertNotification(
                                    notification,
                                    readUrl
                                );

                                updateBadges();
                                deliverTransientNotification(
                                    notification,
                                    readUrl
                                );
                                window.dispatchEvent(
                                    new CustomEvent('adasi:realtime-notification', {
                                        detail: notification,
                                    })
                                );
                                window.AdasiWorkspaceShell?.broadcastNotification?.(notification);
                            }
                        );

                    userChannel.listen(
                        '.negotiation.signal',
                        (signal) => {
                            window.dispatchEvent(
                                new CustomEvent('adasi:negotiation-signal', {
                                    detail: signal,
                                })
                            );
                            window.AdasiWorkspaceShell?.broadcastNegotiationSignal?.(signal);
                        }
                    );

                    const pusherConnection = window.Echo.connector?.pusher?.connection;
                    pusherConnection?.bind?.('state_change', (states) => {
                        const nextState = states?.current || null;
                        publishNegotiationSignalState(nextState === 'connected', nextState);
                    });

                    pusherConnection?.bind?.('error', () => {
                        publishNegotiationSignalState(false, 'error');
                    });

                    const initialConnState = pusherConnection?.state || 'connecting';
                    publishNegotiationSignalState(initialConnState === 'connected', initialConnState);

                    window.addEventListener('adasi:workspace-shell-ready', () => {
                        const current = window.__adasiNegotiationSignalState;
                        if (current) {
                            window.AdasiWorkspaceShell?.broadcastNegotiationSignalState?.(current);
                        }
                    }, { once: true });

                    userChannel.listen(
                        '.export.progress',
                        (progress) => window.AdasiAsyncExport
                            ?.handleProgress?.(progress)
                    );

                } catch (error) {
                    window.AdasiDebug?.error(
                        'Pusher/Echo initialization failed:',
                        error
                    );

                    window.Echo = null;
                    publishNegotiationSignalState(false, 'failed');
                }
            })();
        </script>
    @endif
@endauth

    @stack('scripts')
    @if (!($isWorkspaceEmbed ?? false) && ! isset($exception) && request()->attributes->get('ui.auth_splash_rendered'))
        <template data-auth-splash-layout-ready="app" data-readiness="core"></template>
    @endif
</body>

</html>
