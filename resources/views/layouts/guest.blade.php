<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="js">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="text-scale" content="scale">
        <meta name="color-scheme" content="light dark">
        <style>html[data-theme="dark"],html[data-theme="dark"] body{background-color:#14171B;color-scheme:dark;}</style>
        <script>
            (() => {
                const pref = @js($preferenceFrontendPayload['theme'] ?? 'system');
                const mql = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)');
                const apply = () => {
                    const dark = pref === 'dark' || (pref === 'system' && Boolean(mql && mql.matches));
                    const effective = dark ? 'dark' : 'light';
                    document.documentElement.dataset.theme = effective;
                    const csMeta = document.querySelector?.('meta[name="color-scheme"]');
                    if (csMeta) csMeta.setAttribute('content', effective);
                };
                apply();
                if (pref === 'system' && mql && typeof mql.addEventListener === 'function') {
                    mql.addEventListener('change', apply);
                }
            })();
        </script>
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @include('partials.auth-splash-bootstrap', ['authSplashLayout' => 'guest', 'authSplashReadiness' => 'native-document'])
        @include('partials.i18n-bootstrap')
        <meta name="robots" content="noindex, nofollow">

        <title>ADASI Supplier Portal</title>

        {{-- Favicon --}}
        <link rel="icon" href="{{ asset('assets/images/logo-adasi.png') }}" type="image/png">

        {{-- ADASI Alert --}}
        <link rel="stylesheet" href="{{ asset('assets/css/adasi-alert.css') }}?v={{ filemtime(public_path('assets/css/adasi-alert.css')) }}">

        {{-- Scripts --}}
        @include('partials.loader-logo')
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="tw:font-sans tw:text-on-surface tw:antialiased">
        <a href="#main-content" class="ui-skip-link">{{ __('navigation.skip') }}</a>
        <x-ui.auth-splash :error="isset($exception)" />
        <main id="main-content" tabindex="-1" class="tw:flex tw:min-h-screen tw:flex-col tw:items-center tw:bg-background tw:pt-6 tw:sm:justify-center tw:sm:pt-0">
            <div>
                <a href="/">
                    <x-application-logo class="tw:h-20 tw:w-20 tw:fill-current tw:text-on-surface-variant" />
                </a>
            </div>

            <div class="tw:mt-6 tw:w-full tw:overflow-hidden tw:bg-surface tw:px-6 tw:py-4 tw:shadow-ui-1 tw:sm:max-w-md tw:sm:rounded-ui-md">
                @include('partials.alerts')
                {{ $slot ?? '' }}
                @yield('content')
            </div>
        </main>
        <x-ui.toast-container />
        @if (! isset($exception) && request()->attributes->get('ui.auth_splash_rendered'))
            <template data-auth-splash-layout-ready="guest" data-readiness="native-document"></template>
        @endif
        <script src="{{ asset('assets/js/adasi-alert.js') }}?v={{ filemtime(public_path('assets/js/adasi-alert.js')) }}"></script>
    </body>
</html>
