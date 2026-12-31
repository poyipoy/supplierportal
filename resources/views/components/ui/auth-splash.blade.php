{{-- `template` renders the overlay that the login page shows itself after a correct password (auth-login-splash.js). --}}
@props(['error' => false, 'template' => false])
@php
    $authSplash = $template ? ['reason' => 'post-login'] : request()->attributes->get('ui.auth_splash');
    $authSplashCanRender = $template || ! $error && ! isset($exception)
        && config('ui.auth_splash.enabled', false)
        && request()->attributes->get('ui.auth_splash_bootstrap_available') === true
        && is_array($authSplash)
        && in_array($authSplash['reason'] ?? null, ['login-page', 'post-login', 'post-logout'], true);
    // After sign-in the logo crosses from one page to the next, which only the frame sheet can do (auth-splash.css).
    $authSplashFrames = ($authSplash['reason'] ?? null) === 'post-login';
    $authSplashWebpFile = $authSplashFrames ? 'assets/images/logo-adasi-frames.webp' : 'assets/images/logo-adasi.webp';
    $authSplashWebpVersion = is_file(public_path($authSplashWebpFile)) ? @filemtime(public_path($authSplashWebpFile)) : null;
    $authSplashWebpUrl = asset($authSplashWebpFile).($authSplashWebpVersion ? '?v='.$authSplashWebpVersion : '');
@endphp
@if ($authSplashCanRender)
    @php if (! $template) { request()->attributes->set('ui.auth_splash_rendered', true); } @endphp
    <div class="auth-splash" {{ $template ? 'data-login-splash' : 'data-auth-splash' }} data-splash-reason="{{ $authSplash['reason'] }}" hidden aria-hidden="true">
        <div class="auth-splash__panel" tabindex="-1" aria-describedby="auth-splash-status">
            <div class="auth-splash__brand" aria-hidden="true">
                <picture @class(['auth-splash__picture', 'auth-splash__picture--frames' => $authSplashFrames])>
                    <source
                        media="(prefers-reduced-motion: reduce)"
                        srcset="{{ asset('assets/images/logo-adasi-wordmark.png') }}"
                    >
                    <source
                        type="image/webp"
                        srcset="{{ $authSplashWebpUrl }}"
                    >
                    <img
                        class="auth-splash__media"
                        {{ $template ? 'data-login-splash-media' : 'data-auth-splash-media' }}
                        data-fallback-src="{{ asset('assets/images/logo-adasi-wordmark.png') }}"
                        src="{{ $authSplashFrames ? $authSplashWebpUrl : asset('assets/images/logo-adasi.gif') }}"
                        alt=""
                        width="384"
                        height="153"
                        decoding="async"
                        fetchpriority="low"
                        loading="eager"
                        draggable="false"
                    >
                </picture>
            </div>
            <span id="auth-splash-status" class="auth-splash__sr-only"{{ $template ? '' : ' data-auth-splash-status' }} role="status" aria-live="polite" aria-atomic="true">{{ __('auth.splash.loading') }}</span>
        </div>
        @unless ($template)
            <button class="auth-splash__skip" data-auth-splash-skip type="button" hidden disabled>{{ __('auth.splash.skip') }}</button>
        @endunless
    </div>
@endif
