{{-- Shown by resources/js/auth-login-splash.js after a correct password or code, while the portal page is prepared. --}}
@php
    $loginSplashStyles = \App\Support\Auth\PostLoginHandoff::enabled()
        ? @file_get_contents(resource_path('css/auth-splash.css'))
        : false;
@endphp
@if (is_string($loginSplashStyles))
    <template data-login-splash-template data-portal-assets="{{ json_encode(\App\Support\Auth\PostLoginHandoff::portalAssets(), JSON_UNESCAPED_SLASHES) }}">
        <style>{!! $loginSplashStyles !!}</style>
        <x-ui.auth-splash template />
    </template>
@endif
